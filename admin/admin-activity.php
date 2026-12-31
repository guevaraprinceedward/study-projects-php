<?php

// Load the core feature functions, database connections, and shared utilities.
require_once __DIR__ . '/feat-core.php';

// Define the available system pages and their corresponding display names.
// These labels are used to identify which feature generated each activity.
$PAGES = [

    'admin-staff-tasks.php'   => 'Staff Tasks',
    'admin-shifts.php'        => 'Shift Schedule',
    'admin-cash.php'          => 'Cash Drawer',
    'admin-expenses.php'      => 'Expenses & Purchases',
    'customer-feedback.php'   => 'Customer Form',
    'admin-feedback.php'      => 'Customer Feedback',
    'admin-announcements.php' => 'Announcements',
    'admin-incidents.php'     => 'Incidents & Repairs',
    'admin-permissions.php'   => 'Access Requests'

];

// Retrieve the selected feature filter. The default is "all".
$filter = get_choice('feature', ['all' => 1] + $PAGES, 'all');

// Selected period. By default it starts seven days before today and ends today.
$today = date('Y-m-d');
$from  = get_date('from', date('Y-m-d', strtotime('-7 days')));
$to    = get_date('to', $today);

// Retrieve activities created within the selected date range.
$sql  = 'SELECT * FROM ft_activity WHERE DATE(created_at) BETWEEN ? AND ?';
$args = [$from, $to];

// Narrow down to one feature when selected.
if ($filter !== 'all') {

    $sql   .= ' AND page = ?';
    $args[] = $filter;

}

// Latest 300 records, newest first.
$list = all("$sql ORDER BY id DESC LIMIT 300", $args);

// Prepare the records for the interactive view (display only).
$data = array_map(fn($a) => [

    'id'     => (int) $a['id'],
    'at'     => (string) $a['created_at'],
    'when'   => dt($a['created_at']),
    'actor'  => (string) $a['actor'],
    'role'   => ucwords(str_replace('_', ' ', (string) $a['role'])),
    'page'   => (string) $a['page'],
    'feat'   => $PAGES[$a['page']] ?? (string) $a['page'],
    'detail' => (string) $a['detail']

], $list);

// Quick period links (same GET parameters as the filter form).
$presets = [

    'Today'   => $today,
    '7 days'  => date('Y-m-d', strtotime('-7 days')),
    '30 days' => date('Y-m-d', strtotime('-30 days'))

];

layout_start('Activity Log');
?>
<style>

    /* ══════════════════════════════════════════════════════════════════
       ACTIVITY LOG — control room: 24-hour dial · log · people/features.
       Glass at solid na kulay lang, walang gradient.
       ══════════════════════════════════════════════════════════════════ */
    .al {

        --ink:#f0ead8; 
        --mut:#a6a390; 
        --au:#c9a84c; 
        --au2:#e0c377;
        --ln:rgba(255,255,255,.13); 
        --ln2:rgba(255,255,255,.08);
        --ease:cubic-bezier(.22,1,.36,1);
        position:relative; 
        isolation:isolate;
        display:flex; 
        flex-direction:column; 
        gap:16px;
        width:100%; 
        max-width:1280px; 
        margin:0 auto;
        font-family:'Jost',sans-serif; 
        color:var(--ink)
    
    }

    .al *,.al *::before,.al *::after { 
        
        box-sizing:border-box 
    
    }

    .al [hidden] { 
        
        display:none !important 
    
    }

    .al::before,.al::after { 
        
        content:''; 
        position:absolute; 
        z-index:-1; 
        width:340px; 
        height:340px; 
        border-radius:50%; 
        filter:blur(100px); 
        pointer-events:none 
    
    }

    .al::before { 
        
        top:40px; 
        left:0; 
        background:rgba(201,168,76,.17) 
    
    }

    .al::after { 
        
        bottom:0; 
        right:0; 
        background:rgba(111,168,214,.12) 
    
    }

    .al-glass {

        min-width:0;
        background:rgba(255,255,255,.052);
        border:1px solid var(--ln);
        border-radius:24px;
        box-shadow:0 24px 60px rgba(0,0,0,.34),inset 0 1px 0 rgba(255,255,255,.14);
        -webkit-backdrop-filter:blur(28px) saturate(170%);
        backdrop-filter:blur(28px) saturate(170%)
    
    }

    .al h2,.al h3 { 
        
        margin:0; 
        font-family:'Cormorant Garamond',serif; 
        font-weight:700; 
        color:var(--ink); 
        text-transform:none; 
        letter-spacing:0 
    
    }

    .al h2 { 
        
        font-size:30px; 
        line-height:1.05 
    
    }

    .al h3 { 
            
        font-size:20px 
    
    }

    .al .b { 
        
        display:inline-flex; 
        align-items:center; 
        justify-content:center; 
        gap:6px; 
        width:auto; 
        min-height:36px; 
        margin:0; 
        padding:0 14px; 
        border-radius:11px; 
        border:1px solid var(--ln); 
        background:rgba(255,255,255,.05); 
        color:var(--ink); 
        font:500 12.5px 'Jost',sans-serif; 
        text-transform:none; 
        letter-spacing:0; 
        text-decoration:none; 
        white-space:nowrap; 
        cursor:pointer; 
        transition:background .2s,border-color .2s 
    
    }

    .al .b:hover { 
        
        background:rgba(201,168,76,.15); 
        border-color:rgba(201,168,76,.55) 
    
    }

    .al .b.au { 
        
        background:var(--au); 
        border-color:var(--au); 
        color:#17130a; 
        font-weight:600 
    
    }

    .al :focus-visible { 
        
        outline:2px solid var(--au); 
        outline-offset:2px 
    
    }

    .al input,.al select { 
        
        width:100%; 
        height:36px; 
        margin:0; 
        padding:0 10px; 
        border-radius:11px; 
        border:1px solid var(--ln); 
        background:rgba(0,0,0,.28); 
        color:var(--ink); 
        font:400 12.5px 'Jost',sans-serif; 
        color-scheme:dark 
    
    }

    .al select option { 
        
        background:#1a1a16 
    
    }

    /* ── Command bar ── */
    .al-bar {

        display:flex;
        flex-wrap:wrap;
        align-items:center;
        justify-content:space-between;
        gap:12px 20px;
        padding:14px 20px
    
    }

    .al-bar p {
        
        margin:2px 0 0;
        font-size:12px;
        color:var(--mut)
    
    }

    .al-tools {
        
        display:flex;
        flex-wrap:wrap;
        align-items:flex-end;
        gap:10px
    
    }

    .al-seg {
        
        display:flex;
        gap:3px;
        padding:3px;
        border-radius:13px;
        border:1px solid var(--ln2);
        background:rgba(0,0,0,.26)
    
    }

    .al-seg a {

        padding:6px 13px;
        border-radius:10px;
        color:var(--mut);
        font-size:12px;
        font-weight:500;
        text-decoration:none;
        white-space:nowrap

    }
    .al-seg a[aria-current=true] {

        background:rgba(201,168,76,.22);
        color:var(--au2)

    }

    .al form.al-form {

        display:flex;
        flex-direction:row;
        flex-wrap:wrap;
        align-items:flex-end;
        gap:8px;
        margin:0

    }

    .al-form label {

        display:block;
        margin:0;
        font:400 9.5px 'Jost',sans-serif;
        letter-spacing:.15em;
        text-transform:uppercase;
        color:var(--mut)

    }

    .al-form label > * {

        display:block;
        margin-top:3px

    }

    .al-form select {

        width:170px

    }

    .al-form input {

        width:138px

    }

    /* ── Tatlong column ── */
    .al-main {

        display:grid;
        grid-template-columns:minmax(260px,300px) minmax(0,1fr) minmax(230px,270px);
        gap:16px;
        height:700px

    }

    .al-left {

        display:flex;
        flex-direction:column;
        min-height:0;
        overflow-y:auto;
        padding:16px;
        scrollbar-width:thin

    }

    .al-left > * {

        flex:none

    }
    
    .al-hd {
        
        display:flex;
        align-items:baseline;
        justify-content:space-between;
        gap:8px
    
    }

    .al-hd small {
        
        font-size:11px;
        color:var(--mut)
    
    }

    .al-left > svg {
        
        width:100%;
        height:270px;
        margin:6px 0 10px;
        overflow:visible
    
    }

    .al-byday {
        
        display:flex;
        flex-direction:column;
        height:150px;
        margin-bottom:10px;
        overflow:hidden
    
    }

    .al-byday > small {
        
        font-size:9.5px;
        letter-spacing:.14em;
        text-transform:uppercase;
        color:var(--mut)
    
    }

    .al-days {
        
        flex:1;
        min-height:0;
        display:flex;
        align-items:stretch;
        gap:4px;
        margin-top:6px
    
    }

    .al .al-day {
        
        flex:1;
        display:flex;
        flex-direction:column;
        align-items:center;
        justify-content:flex-end;
        gap:3px;
        min-width:0;
        margin:0;
        padding:0;
        border:0;
        border-radius:8px;
        background:none;
        color:var(--mut);
        font:400 9.5px 'Jost',sans-serif;
        cursor:pointer
    
    }

    .al .al-day:hover {
        
        background:rgba(255,255,255,.06)
    
    }

    .al .al-day[aria-pressed=true] {
        
        background:rgba(201,168,76,.18);
        color:var(--au2)
    
    }

    .al-day span {
        
        flex:1;
        min-height:0;
        display:flex;
        align-items:flex-end;
        justify-content:center;
        width:100%
    
    }
    
    .al-day i {

        display:block;
        width:min(16px,70%);
        border-radius:4px 4px 0 0;
        background:var(--au)
    
    }

    .al.fit .al-left > svg {
        
        flex:0 1 270px;
        min-height:150px
    
    }

    .al.fit .al-byday {
        
        flex:1 0 84px;
        height:84px
    
    }

    .al-slot {
        
        cursor:pointer;
        outline:none
    
    }

    .al-slot .bg {
        
        fill:rgba(255,255,255,.055);
        transition:fill .2s
    
    }

    .al-slot .fg {
        
        fill:var(--au);
        transition:fill .2s
    
    }
    
    .al-slot:hover .bg,.al-slot:focus-visible .bg {
        
        fill:rgba(255,255,255,.15)
    
    }

    .al-slot[aria-pressed=true] .bg {
        
        fill:rgba(201,168,76,.28)
    
    }

    .al-slot[aria-pressed=true] .fg {
        
        fill:var(--ink)
    
    }

    .al svg text {

        fill:var(--mut);
        font:400 10px 'Jost',sans-serif

    }

    .al svg text.big {

        fill:var(--ink);
        font:700 36px 'Cormorant Garamond',serif;
        font-variant-numeric:lining-nums
    
    }

    .al-tiles {
        
        display:grid;
        grid-template-columns:1fr 1fr;
        gap:8px;
        margin-top:auto
    
    }

    .al-tile {
        
        min-width:0;
        padding:9px 12px;
        border-radius:14px;
        border:1px solid var(--ln2);
        background:rgba(0,0,0,.22)
    
    }

    .al-tile small {

        display:block;
        font-size:9.5px;
        letter-spacing:.14em;
        text-transform:uppercase;
        color:var(--mut)

    }

    .al-tile b {

        display:block;
        overflow:hidden;
        text-overflow:ellipsis;
        white-space:nowrap;
        font:700 23px/1.25 'Cormorant Garamond',serif;
        font-variant-numeric:lining-nums

    }

    /* ── Log ── */
    .al-log {

        display:flex;
        flex-direction:column;
        min-height:0;
        overflow:hidden;
        container-type:inline-size
    
    }

    .al-lhd {
        
        display:flex;
        flex-wrap:wrap;
        align-items:center;
        gap:8px;
        padding:12px 14px
    
    }

    .al-lhd input {
        
        flex:1;
        width:auto;
        min-width:140px
    
    }

    .al-lhd select {
        
        width:130px
    
    }

    .al-chips {
        
        display:flex;
        flex-wrap:wrap;
        gap:6px;
        padding:0 14px 10px
    
    }

    .al .al-chips button {
        
        margin:0;
        padding:3px 11px;
        border-radius:20px;
        border:1px solid var(--au);
        background:rgba(201,168,76,.14);
        color:var(--au2);
        font:500 11px 'Jost',sans-serif;
        cursor:pointer
    
    }
    
    .al-cols,.al .al-row {
        
        display:grid;
        grid-template-columns:74px minmax(0,1fr) minmax(0,.9fr) minmax(0,1.7fr);
        align-items:center;
        gap:12px;
        padding:0 16px
    
    }

    .al-cols {
        
        padding-top:8px;
        padding-bottom:8px;
        border-block:1px solid var(--ln2);
        background:rgba(0,0,0,.3);
        font-size:9.5px;
        letter-spacing:.16em;
        text-transform:uppercase;
        color:var(--au2)
    
    }

    .al-rows {
        
        flex:1;
        min-height:0;
        overflow-y:auto;
        scrollbar-width:thin;
        scrollbar-color:rgba(201,168,76,.35) transparent
    
    }

    .al .al-row {
        
        width:100%;
        min-height:56px;
        margin:0;
        padding-top:8px;
        padding-bottom:8px;
        border:0;
        border-bottom:1px solid var(--ln2);
        border-radius:0;
        background:none;
        color:var(--ink);
        font:400 12.5px 'Jost',sans-serif;
        text-align:left;
        text-transform:none;
        letter-spacing:0;
        cursor:pointer;
        transition:background .2s,box-shadow .2s
    
    }
    
    .al .al-row:hover {
        
        background:rgba(255,255,255,.06);
        box-shadow:inset 3px 0 0 var(--au)
    
    }

    .al-row time {
        
        font-variant-numeric:tabular-nums;
        line-height:1.3
    
    }

    .al-row time small,.al-who small {
        
        display:block;
        font-size:10.5px;
        color:var(--mut)
    
    }

    .al-who {
        
        display:flex;
        align-items:center;
        gap:9px;
        min-width:0
    
    }

    .al-who > span:last-child {
        
        min-width:0
    
    }

    .al-who strong {
        
        display:block;
        overflow:hidden;
        text-overflow:ellipsis;
        white-space:nowrap;
        font-weight:500
    
    }

    .al-av {

        flex:none;
        display:inline-flex;
        align-items:center;
        justify-content:center;
        width:30px;
        height:30px;
        border-radius:10px;
        border:1px solid var(--c);
        color:var(--c);
        background:rgba(0,0,0,.25);
        font-size:11px;
        font-weight:600

    }

    .al-feat {

        display:flex;
        align-items:center;
        gap:7px;
        min-width:0;
        font-size:11.5px
        
    }

    .al-feat i {

        flex:none;
        width:8px;
        height:8px;
        border-radius:3px;
        background:var(--c)

    }

    .al-feat span {
        
        overflow:hidden;
        text-overflow:ellipsis;
        white-space:nowrap
    
    }

    .al-what {
        
        display:-webkit-box;
        -webkit-line-clamp:2;
        -webkit-box-orient:vertical;
        overflow:hidden;
        overflow-wrap:anywhere;
        line-height:1.4
    
    }

    .al-foot {
        
        display:flex;
        align-items:center;
        justify-content:space-between;
        flex-wrap:wrap;
        gap:8px;
        padding:9px 14px;
        border-top:1px solid var(--ln2);
        font-size:11.5px;
        color:var(--mut)
    
    }

    .al-pg {
        
        display:flex;
        align-items:center;
        gap:8px
    
    }

    .al .al-pg .b {
        
        min-height:30px;
        padding:0 11px
    
    }

    .al .b:disabled {
        
        opacity:.35;
        cursor:default
    
    }

    .al-nil {
        
        display:flex;
        flex-direction:column;
        align-items:center;
        justify-content:center;
        height:100%;
        min-height:220px;
        padding:20px;
        text-align:center;
        font-size:12.5px;
        color:var(--mut)
    
    }

    .al-nil b {
        
        margin-bottom:4px;
        font:700 25px 'Cormorant Garamond',serif;
        color:var(--ink)
    
    }

    @container (max-width:620px) {

        .al-cols {
            
            display:none
        
        }
        
        .al .al-row {
            
            grid-template-columns:62px minmax(0,1fr) minmax(0,1fr);
            gap:5px 10px
        
        }

        .al-row time {
            
            grid-row:1 / span 2
        
        }

        .al-what {
            
            grid-column:2 / -1
        
        }

    }

    /* ── People + features ── */
    .al-right {

        display:grid;
        grid-template-rows:minmax(0,1fr) minmax(0,1fr);
        gap:16px;
        min-height:0;
        min-width:0

    }

    .al-rank {

        display:flex;
        flex-direction:column;
        min-height:0;
        padding:14px 12px 10px

    }

    .al-rank .al-hd {

        padding:0 4px 8px
    
    }

    .al-list {
        
        flex:1;
        min-height:0;
        overflow-y:auto;
        display:flex;
        flex-direction:column;
        gap:5px;
        scrollbar-width:thin
    
    }

    .al .al-item {
        
        flex:none;
        display:grid;
        grid-template-columns:auto minmax(0,1fr) auto;
        align-items:center;
        gap:3px 10px;
        width:100%;
        margin:0;
        padding:7px 10px;
        border-radius:13px;
        border:1px solid transparent;
        background:rgba(0,0,0,.18);
        color:var(--ink);
        font:400 12.5px 'Jost',sans-serif;
        text-align:left;
        text-transform:none;
        letter-spacing:0;
        cursor:pointer
    
    }

    .al .al-item:hover {
        
        border-color:var(--ln)
    
    }

    .al .al-item[aria-pressed=true] {
        
        border-color:var(--au);
        background:rgba(201,168,76,.15)
    
    }

    .al-item > :first-child {
        
        grid-row:1 / span 2
    }

    .al-item > i {
        
        width:9px;
        height:100%;
        min-height:22px;
        border-radius:4px;
        background:var(--c)

    }

    .al-item > span:nth-child(2) {
        
        overflow:hidden;
        text-overflow:ellipsis;
        white-space:nowrap
    
    }

    .al-item > em {
        
        font-style:normal;
        font-size:11.5px;
        color:var(--mut)
    
    }

    .al-item > u {
        
        grid-column:2 / -1;
        height:3px;
        border-radius:3px;
        background:rgba(255,255,255,.08);
        overflow:hidden;
        text-decoration:none
    
    }

    .al-item > u b {
        
        display:block;
        height:100%;
        background:var(--c)
    
    }

    .al-list p {
        
        margin:20px 0;
        text-align:center;
        font-size:12px;
        color:var(--mut)
    
    }

    /* ── Sakto sa espasyo sa ilalim ng topbar ── */
    .al.fit .al-bar {
        
        flex:none
    
    }

    .al.fit .al-main {
        
        flex:1;
        height:auto;
        min-height:0;
        grid-template-rows:minmax(0,1fr)
    
    }

    @media(max-width:1180px) {

        .al-main {
            
            grid-template-columns:1fr 1fr;
            height:auto
        
        }

        .al-log {
           
            grid-column:1 / -1;
            grid-row:1;
            height:620px
        
        }

        .al-right {
            
            grid-template-rows:auto auto
        
        }

        .al-list {
            
            max-height:240px
        
        }

    }

    @media(max-width:700px) {
        
        .al-main {
            
            grid-template-columns:minmax(0,1fr)
        
        }

        .al-tools,.al form.al-form {
            
            width:100%
        
        }

        .al-form label {
            
            flex:1 1 130px
        
        }

        .al-form select,.al-form input {
            
            width:100%
        
        }

    }

    /* ── Modal (nasa body) ── */
    .alx {

        position:fixed;
        inset:0;
        z-index:100000;
        display:flex;
        align-items:center;
        justify-content:center;
        padding:18px;
        background:rgba(5,5,4,.66);
        -webkit-backdrop-filter:blur(8px);
        backdrop-filter:blur(8px);
        font-family:'Jost',sans-serif;
        color:#f0ead8

    }

    .alx[hidden] {
        
        display:none
    
    }

    .alx * {

        box-sizing:border-box
    
    }

    .alx-box {
        
        width:min(470px,100%);
        max-height:100%;
        overflow-y:auto;
        padding:22px;
        border-radius:26px;
        border:1px solid rgba(255,255,255,.16);
        background:rgba(34,33,26,.88);
        box-shadow:0 40px 90px rgba(0,0,0,.6),inset 0 1px 0 rgba(255,255,255,.15)
    
    }

    .alx-hd {
        
        display:flex;
        align-items:center;
        gap:13px
    
    }

    .alx-hd > div {
        
        flex:1;
        min-width:0
    
    }
    
    .alx h3 {
        
        margin:0;
        font:700 26px/1.1 'Cormorant Garamond',serif;
        color:#f0ead8;
        overflow-wrap:anywhere
    
    }

    .alx small {
        
        font-size:12px;
        color:#a6a390
    
    }

    .alx .al-av {

        display:inline-flex;
        align-items:center;
        justify-content:center;
        flex:none;
        width:46px;
        height:46px;
        border-radius:15px;
        border:1px solid var(--c);
        color:var(--c);
        font-weight:600
    
    }

    .alx p {
        
        margin:16px 0;
        padding:14px 16px;
        border-radius:16px;
        border:1px solid rgba(255,255,255,.08);
        background:rgba(0,0,0,.28);
        font-size:14px;
        line-height:1.55;
        white-space:pre-wrap;
        overflow-wrap:anywhere
    
    }

    .alx dl {
        
        display:grid;
        grid-template-columns:90px minmax(0,1fr);
        gap:8px 12px;
        margin:0;
        font-size:13px
    
    }

    .alx dt {
        
        color:#a6a390;
        font-weight:400
    
    }

    .alx dd {
        
        margin:0
    
    }

    .alx-ft {
        
        display:flex;
        flex-wrap:wrap;
        gap:8px;
        margin-top:18px
    
    }

    .alx button {

        width:auto;
        margin:0;
        min-height:38px;
        padding:0 14px;
        border-radius:12px;
        border:1px solid rgba(255,255,255,.14);
        background:rgba(255,255,255,.06);
        color:#f0ead8;
        font:500 12.5px 'Jost',sans-serif;
        cursor:pointer
    
    }

    .alx button:hover {
        
        border-color:#c9a84c
    
    }

    .alx button:disabled {
        
        opacity:.35;
        cursor:default
    
    }

    .alx button.au {
        
        flex:1;
        background:#c9a84c;
        border-color:#c9a84c;
        color:#17130a;
        font-weight:600
    
    }

    .al-print {
        
        display:none
    
    }

    @media(prefers-reduced-motion:reduce) {

        .al * {
            
            transition:none !important
        
        }

    }

    @media print {
        
        #sidebar,.sidebar,.topbar,.al-screen,.alx {
            
            display:none !important
        
        }

        html,body,.main,.content {
            
            background:#fff !important;
            margin:0 !important;
            padding:0 !important
        
        }

        .al,.al.fit {
            
            display:block;
            width:100% !important;
            max-width:none !important;
            height:auto !important;
            margin:0 !important;
            color:#000
        
        }

        .al::before,.al::after {
            
            display:none
        
        }

        .al-print {
            
            display:block
        
        }

        .al-print h1 {
            
            margin:0 0 8px;
            font:700 20px 'Cormorant Garamond',serif;
            color:#000
        
        }

        .al-print table {
            
            width:100%;
            border-collapse:collapse;
            font-size:10.5px
        
        }

        .al-print th,.al-print td {
            
            border:1px solid #999;
            padding:4px 6px;
            text-align:left;
            color:#000
        
        }

        .al-print tr {
            
            break-inside:avoid
        
        }
        
    }

</style>

<div class="al" id="al">

    <header class="al-screen al-glass al-bar">
        <div>
            <h2>Who did what</h2>
            <p><?= e(date('M j, Y', strtotime($from)) . ($from === $to ? '' : ' – ' . date('M j, Y', strtotime($to)))) ?> · <?= e($filter === 'all' ? 'All features' : $PAGES[$filter]) ?></p>
        </div>
        <div class="al-tools">
            <nav class="al-seg" aria-label="Quick period">
                <?php foreach ($presets as $label => $start): ?>
                    <a href="?<?= e(http_build_query(['feature' => $filter, 'from' => $start, 'to' => $today])) ?>" aria-current="<?= $from === $start && $to === $today ? 'true' : 'false' ?>"><?= e($label) ?></a>
                <?php endforeach; ?>
            </nav>
            <form class="al-form" method="get">
                <label>Feature
                    <select name="feature">
                        <?php foreach (['all' => 'All features'] + $PAGES as $k => $v): ?>
                            <option value="<?= e($k) ?>" <?= $filter === $k ? 'selected' : '' ?>><?= e($v) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>From <input type="date" name="from" value="<?= e($from) ?>"></label>
                <label>To <input type="date" name="to" value="<?= e($to) ?>"></label>
                <button class="b au">View</button>
            </form>
        </div>
    </header>

    <div class="al-screen al-main">

        <section class="al-glass al-left">
            <div class="al-hd"><h3>24-hour dial</h3><small>click an hour</small></div>
            <svg id="dial" viewBox="0 0 300 300" role="group" aria-label="Activities per hour of the day"></svg>
            <div class="al-byday"><small>By day · click to filter</small><div class="al-days" id="byday"></div></div>
            <div class="al-tiles" id="tiles"></div>
        </section>

        <section class="al-glass al-log">
            <div class="al-lhd">
                <input type="search" id="q" placeholder="Search name, action or feature…" aria-label="Search" autocomplete="off">
                <select id="sort" aria-label="Sort"><option value="new">Newest first</option><option value="old">Oldest first</option></select>
                <button type="button" class="b" id="csv">CSV</button>
                <button type="button" class="b" onclick="window.print()">Print</button>
            </div>
            <div class="al-chips" id="chips" hidden></div>
            <div class="al-cols" aria-hidden="true"><span>When</span><span>Who</span><span>Feature</span><span>What happened</span></div>
            <div class="al-rows" id="rows"></div>
            <div class="al-foot">
                <span id="count"></span>
                <span class="al-pg">
                    <button type="button" class="b" data-pg="-1" aria-label="Previous page">‹</button>
                    <span id="pageTxt"></span>
                    <button type="button" class="b" data-pg="1" aria-label="Next page">›</button>
                </span>
            </div>
        </section>

        <div class="al-right">
            <section class="al-glass al-rank">
                <div class="al-hd"><h3>People</h3><small id="nPeople"></small></div>
                <div class="al-list" id="people"></div>
            </section>
            <section class="al-glass al-rank">
                <div class="al-hd"><h3>Features</h3><small id="nFeats"></small></div>
                <div class="al-list" id="feats"></div>
            </section>
        </div>

    </div>

    <div class="al-print" id="print"></div>

    <div class="alx" id="modal" hidden><div class="alx-box" id="box" role="dialog" aria-modal="true" aria-labelledby="alTitle"></div></div>

</div>

<script>

(function () {

    const ALL = <?= json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
    const PAGES = <?= json_encode(array_keys($PAGES), JSON_HEX_TAG) ?>;
    const PERIOD = <?= json_encode("$from to $to", JSON_HEX_TAG) ?>;
    const PER = 25;
    const COLORS = ['#c9a84c', '#7cbc64', '#6fa8d6', '#e0952f', '#e86a6a', '#b79ae0', '#5fc2b0', '#d98ab0', '#b8b49c'];

    const $ = s => document.querySelector(s);
    const esc = s => String(s).replace(/[&<>"']/g, c => `&#${c.charCodeAt(0)};`);
    const root = $('#al'), modal = $('#modal');
    const F = { day: null, hour: null, actor: null, page: null, q: '', sort: 'new' };
    let page = 1, openId = null, lastFocus = null;

    const hourOf = a => +a.at.slice(11, 13);
    const dayOf = a => a.at.slice(0, 10);
    const fmtDay = k => new Date(k + 'T12:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
    const fmtTime = a => { const h = hourOf(a); return `${h % 12 || 12}:${a.at.slice(14, 16)} ${h < 12 ? 'AM' : 'PM'}`; };
    const hourName = h => `${h % 12 || 12} ${h < 12 ? 'AM' : 'PM'}`;
    const initials = n => n.split(/[\s_.]+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase() || '?';
    const featColor = p => COLORS[Math.max(0, PAGES.indexOf(p)) % COLORS.length];
    const actorColor = n => COLORS[[...n].reduce((t, c) => t + c.charCodeAt(0), 0) % COLORS.length];

    /* mga record na pasado sa filters; "skip" = huwag isama ang sariling filter ng panel */
    function filtered(skip) {

        return ALL.filter(a =>
            (skip === 'day' || F.day === null || dayOf(a) === F.day) &&
            (skip === 'hour' || F.hour === null || hourOf(a) === F.hour) &&
            (skip === 'actor' || F.actor === null || a.actor === F.actor) &&
            (skip === 'page' || F.page === null || a.page === F.page) &&
            (!F.q || `${a.actor} ${a.role} ${a.feat} ${a.detail}`.toLowerCase().includes(F.q)));

    }

    const shown = () => { const l = filtered(); return F.sort === 'old' ? l.reverse() : l; };

    const tally = (list, key) => {

        const m = new Map();

        list.forEach(a => m.set(key(a), (m.get(key(a)) || 0) + 1));

        return [...m].sort((a, b) => b[1] - a[1]);

    };

    function wedge(i, r1, r2) {

        const at = (deg, r) => { const t = (deg - 90) * Math.PI / 180; return `${(150 + r * Math.cos(t)).toFixed(2)} ${(150 + r * Math.sin(t)).toFixed(2)}`; };
        const a = i * 15 + 1.2, b = i * 15 + 13.8;

        return `M${at(a, r1)}L${at(a, r2)}A${r2} ${r2} 0 0 1 ${at(b, r2)}L${at(b, r1)}A${r1} ${r1} 0 0 0 ${at(a, r1)}Z`;

    }

    function renderDial() {

        const hours = Array(24).fill(0);

        filtered('hour').forEach(a => hours[hourOf(a)]++);

        const max = Math.max(1, ...hours), svg = $('#dial');
        const focused = svg.contains(document.activeElement) ? document.activeElement.dataset.hour : null;

        svg.innerHTML = hours.map((n, h) => `
            <g class="al-slot" data-hour="${h}" tabindex="0" role="button" aria-pressed="${F.hour === h}" aria-label="${hourName(h)}: ${n} activities">
                <title>${hourName(h)} · ${n} activit${n === 1 ? 'y' : 'ies'}</title>
                <path class="bg" d="${wedge(h, 58, 128)}"/>
                ${n ? `<path class="fg" d="${wedge(h, 58, 58 + Math.max(7, n / max * 70))}"/>` : ''}
            </g>`).join('') +
            `<text x="150" y="13" text-anchor="middle">12 AM</text><text x="287" y="154" text-anchor="middle">6 AM</text>
             <text x="150" y="296" text-anchor="middle">12 PM</text><text x="13" y="154" text-anchor="middle">6 PM</text>
             <text class="big" x="150" y="156" text-anchor="middle">${F.hour === null ? filtered().length : hours[F.hour]}</text>
             <text x="150" y="175" text-anchor="middle">${F.hour === null ? 'activities' : 'at ' + hourName(F.hour)}</text>`;

        if (focused !== null) svg.querySelector(`[data-hour="${focused}"]`)?.focus();

    }

    function renderTiles() {

        const list = filtered();
        const peak = tally(list, hourOf)[0], day = tally(list, dayOf)[0];

        $('#tiles').innerHTML = [

            ['Activities', list.length],
            ['People involved', new Set(list.map(a => a.actor)).size],
            ['Peak hour', peak ? hourName(peak[0]) : '—'],
            ['Busiest day', day ? fmtDay(day[0]) : '—']
        
        ].map(([l, v]) => `<div class="al-tile"><small>${l}</small><b>${v}</b></div>`).join('');

    }

    function renderDays() {

        const box = $('#byday'), focused = box.contains(document.activeElement) ? document.activeElement.dataset.day : null;
        const days = tally(filtered('day'), dayOf).sort((a, b) => a[0].localeCompare(b[0])).slice(-14);
        const max = Math.max(1, ...days.map(d => d[1]));

        box.innerHTML = days.map(([k, n]) => `
            <button type="button" class="al-day" data-day="${k}" aria-pressed="${F.day === k}" title="${fmtDay(k)} · ${n}" aria-label="${fmtDay(k)}: ${n} activities">
                <span><i style="height:${Math.max(6, n / max * 100)}%"></i></span>${+k.slice(8)}
            </button>`).join('');

        if (focused) 
            
            box.querySelector(`[data-day="${focused}"]`)?.focus();

    }

    function renderRanks() {

        const draw = (box, rows, html) => {

            const focused = box.contains(document.activeElement) ? document.activeElement.dataset.val : null;

            box.innerHTML = rows.map(html).join('') || '<p>Nothing here yet.</p>';

            if (focused !== null) [...box.querySelectorAll('[data-val]')].find(b => b.dataset.val === focused)?.focus();

        };

        const people = tally(filtered('actor'), a => a.actor), feats = tally(filtered('page'), a => a.page);

        draw($('#people'), people, ([name, n]) => `
            <button type="button" class="al-item" data-f="actor" data-val="${esc(name)}" aria-pressed="${F.actor === name}" style="--c:${actorColor(name)}">
                <span class="al-av">${esc(initials(name))}</span><span>${esc(name)}</span><em>${n}</em><u><b style="width:${n / people[0][1] * 100}%"></b></u>
            </button>`);

        draw($('#feats'), feats, ([p, n]) => `
            <button type="button" class="al-item" data-f="page" data-val="${esc(p)}" aria-pressed="${F.page === p}" style="--c:${featColor(p)}">
                <i></i><span>${esc(ALL.find(a => a.page === p).feat)}</span><em>${n}</em><u><b style="width:${n / feats[0][1] * 100}%"></b></u>
            </button>`);

        $('#nPeople').textContent = people.length || '';
        $('#nFeats').textContent = feats.length || '';

    }

    function renderRows() {

        const list = shown(), pages = Math.max(1, Math.ceil(list.length / PER));

        page = Math.min(Math.max(1, page), pages);

        const today = new Date().toLocaleDateString('en-CA');

        $('#rows').innerHTML = list.slice((page - 1) * PER, page * PER).map(a => `
            <button type="button" class="al-row" data-id="${a.id}">
                <time datetime="${esc(a.at)}">${fmtTime(a)}<small>${dayOf(a) === today ? 'Today' : fmtDay(dayOf(a))}</small></time>
                <span class="al-who"><span class="al-av" style="--c:${actorColor(a.actor)}">${esc(initials(a.actor))}</span><span><strong>${esc(a.actor)}</strong><small>${esc(a.role)}</small></span></span>
                <span class="al-feat" style="--c:${featColor(a.page)}"><i></i><span>${esc(a.feat)}</span></span>
                <span class="al-what">${esc(a.detail)}</span>
            </button>`).join('') || `<div class="al-nil"><b>Quiet in here</b>${ALL.length ? 'Nothing matches your filters.' : 'No activity in this period.'}</div>`;

        $('#count').textContent = `${list.length} record${list.length === 1 ? '' : 's'}${ALL.length >= 300 ? ' · latest 300 only' : ''}`;
        $('#pageTxt').textContent = `${page} / ${pages}`;
        $('[data-pg="-1"]').disabled = page <= 1;
        $('[data-pg="1"]').disabled = page >= pages;

        const chips = [

            F.day !== null && ['day', fmtDay(F.day)],
            F.hour !== null && ['hour', hourName(F.hour)],
            F.actor !== null && ['actor', F.actor],
            F.page !== null && ['page', ALL.find(a => a.page === F.page)?.feat || F.page]
        
        ].filter(Boolean);

        $('#chips').hidden = !chips.length;
        $('#chips').innerHTML = chips.map(([k, l]) => `<button type="button" data-clear="${k}" aria-label="Remove filter ${esc(l)}">${esc(l)} ✕</button>`).join('');

        $('#print').innerHTML = `<h1>SIPPERÉ Café — Activity Log · ${esc(PERIOD)}</h1>
            <table><tr><th>When</th><th>Who</th><th>Role</th><th>Feature</th><th>What happened</th></tr>
            ${list.map(a => `<tr><td>${esc(a.when)}</td><td>${esc(a.actor)}</td><td>${esc(a.role)}</td><td>${esc(a.feat)}</td><td>${esc(a.detail)}</td></tr>`).join('') || '<tr><td colspan="5">No activity.</td></tr>'}</table>`;

        $('#csv').disabled = !list.length;

    }

    function renderAll() {

        renderDial();
        renderDays();
        renderTiles();
        renderRanks();
        renderRows();

    }

    function setFilter(key, val) {

        F[key] = val;
        page = 1;
        renderAll();
        $('#rows').scrollTop = 0;

    }

    function renderModal() {

        const list = shown(), i = list.findIndex(a => a.id === openId), a = list[i];

        if (!a) 
            
            return closeModal();

        $('#box').innerHTML = `
            <div class="alx-hd">
                <span class="al-av" style="--c:${actorColor(a.actor)}">${esc(initials(a.actor))}</span>
                <div><h3 id="alTitle">${esc(a.actor)}</h3><small>${esc(a.role)}</small></div>
                <button type="button" data-m="close" aria-label="Close">✕</button>
            </div>
            <p>${esc(a.detail)}</p>
            <dl><dt>Feature</dt><dd>${esc(a.feat)}</dd><dt>When</dt><dd>${esc(a.when)}</dd><dt>Record</dt><dd>#${a.id}</dd></dl>
            <div class="alx-ft">
                <button type="button" data-m="-1" aria-label="Previous record" ${i > 0 ? '' : 'disabled'}>‹</button>
                <button type="button" data-m="1" aria-label="Next record" ${i < list.length - 1 ? '' : 'disabled'}>›</button>
                <button type="button" class="au" data-m="person">All from this person</button>
            </div>`;

    }

    function closeModal() {

        modal.hidden = true;
        openId = null;

        if (lastFocus?.isConnected) 
            
            lastFocus.focus();

    }

    document.body.appendChild(modal);

    document.addEventListener('click', e => {

        const t = e.target;

        if (!modal.hidden) {

            const m = t.closest('[data-m]')?.dataset.m;

            if (t === modal || m === 'close') 
                
                return closeModal();

            if (m === 'person') { 
                
                const a = ALL.find(x => x.id === openId); 
                
                closeModal(); 
                
                return setFilter('actor', a.actor); 
            
            }

            if (m) { 
                
                const list = shown(); 
                
                openId = list[list.findIndex(a => a.id === openId) + +m].id; 
                
                renderModal(); 
            
            }

            return;

        }

        const row = t.closest('.al-row');

        if (row) { 
            
            lastFocus = row; 
            
            openId = +row.dataset.id; 
            
            modal.hidden = false; 
            
            renderModal(); 
            
            return $('[data-m=close]').focus(); 
        
        }

        const hour = t.closest('[data-hour]');

        if (hour) 
            
            return setFilter('hour', F.hour === +hour.dataset.hour ? null : +hour.dataset.hour);

        const day = t.closest('[data-day]');

        if (day) 
            
            return setFilter('day', F.day === day.dataset.day ? null : day.dataset.day);

        const item = t.closest('.al-item');

        if (item) 
            
            return setFilter(item.dataset.f, F[item.dataset.f] === item.dataset.val ? null : item.dataset.val);

        const clear = t.closest('[data-clear]');

        if (clear) 
            
            return setFilter(clear.dataset.clear, null);

        const pg = t.closest('[data-pg]');

        if (pg) { 
            
            page += +pg.dataset.pg; 
            
            renderRows(); 
            
            $('#rows').scrollTop = 0; 
        
        }

    }

    );

    document.addEventListener('keydown', e => {

        if (!modal.hidden) {

            if (e.key === 'Escape') 
                
                closeModal();

            if (e.key === 'Tab') {

                const f = [...modal.querySelectorAll('button:not(:disabled)')], at = f.indexOf(document.activeElement);

                e.preventDefault();
                f[(at + (e.shiftKey ? -1 : 1) + f.length) % f.length]?.focus();

            }

            return;

        }

        const hour = e.target.closest?.('[data-hour]');

        if (hour && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); setFilter('hour', F.hour === +hour.dataset.hour ? null : +hour.dataset.hour); }

    });

    $('#q').addEventListener('input', e => setFilter('q', e.target.value.trim().toLowerCase()));
    $('#sort').addEventListener('change', e => setFilter('sort', e.target.value));

    $('#csv').addEventListener('click', () => {

        const cell = v => `"${String(v).replace(/^[=+\-@\t\r]/, "'$&").replace(/"/g, '""')}"`;

        const lines = [ ['Date', 'Who', 'Role', 'Feature', 'What happened'], ...shown().map(a => [a.at, a.actor, a.role, a.feat, a.detail])];

        const url = URL.createObjectURL(new Blob(['\uFEFF' + lines.map(l => l.map(cell).join(',')).join('\r\n')], { type: 'text/csv;charset=utf-8' }));

        const link = Object.assign(document.createElement('a'), { href: url, download: `activity-log-${PERIOD.replace(/ /g, '-')}.csv` });

        link.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);

    }

    );

    /* sakto ang laki sa espasyo sa tabi ng sidebar at ilalim ng topbar */
    const holder = root.parentElement, holderPad = holder.style.paddingBottom;

    function fit() {

        const side = (document.getElementById('sidebar') || document.querySelector('.sidebar'))?.getBoundingClientRect();

        const left = side && side.right > 0 && side.right < innerWidth / 2 ? side.right : 0;
        const right = document.documentElement.clientWidth;
        const put = (k, v) => root.style.setProperty(k, v, 'important');

        if (side) {

            put('width', Math.min(1800, right - left - (right - left > 700 ? 56 : 24)) + 'px');
            put('max-width', 'none');
            put('margin-left', '0px');
            put('margin-right', '0px');

            const r = root.getBoundingClientRect();

            put('margin-left', (left + right - r.left - r.right) / 2 + 'px');

        }

        const space = innerHeight - (root.getBoundingClientRect().top + scrollY) - 20;
        const fixed = innerWidth > 1180 && right - left > 900 && space >= 540;

        root.classList.toggle('fit', fixed);
        holder.style.paddingBottom = fixed ? '0px' : holderPad;

        if (fixed) 
            
            put('height', space + 'px');
            
        else root.style.removeProperty('height');

    }

    renderAll();
    fit();
    addEventListener('resize', fit);
    addEventListener('load', fit);
    document.fonts?.ready.then(fit);

}

)

();

</script>
<?php

// Finalize the page layout and render the completed interface.
layout_end();